<?php

declare(strict_types=1);

/*
 * A starting chart for Egyptian companies. Have an accountant review it before use.
 */
return [
    ['code' => '1000', 'name' => ['en' => 'Assets', 'ar' => 'الأصول'], 'type' => 'asset', 'children' => [
        ['code' => '1100', 'name' => ['en' => 'Cash and cash equivalents', 'ar' => 'النقدية وما في حكمها'], 'children' => [
            ['code' => '1101', 'name' => ['en' => 'Main cash', 'ar' => 'الخزينة الرئيسية'], 'monetary' => true, 'role' => 'main_cash'],
            ['code' => '1102', 'name' => ['en' => 'Petty cash', 'ar' => 'العهدة النقدية'], 'monetary' => true, 'role' => 'petty_cash'],
            ['code' => '1110', 'name' => ['en' => 'Main bank', 'ar' => 'البنك الرئيسي'], 'monetary' => true, 'role' => 'main_bank'],
            ['code' => '1190', 'name' => ['en' => 'Cash in transit', 'ar' => 'نقدية بالطريق'], 'monetary' => true, 'role' => 'cash_in_transit'],
        ]],
        ['code' => '1200', 'name' => ['en' => 'Receivables', 'ar' => 'المدينون'], 'children' => [
            ['code' => '1201', 'name' => ['en' => 'Accounts receivable', 'ar' => 'العملاء'], 'control' => true, 'monetary' => true, 'role' => 'accounts_receivable'],
            ['code' => '1210', 'name' => ['en' => 'Cheques under collection', 'ar' => 'شيكات تحت التحصيل'], 'monetary' => true, 'role' => 'notes_receivable'],
            ['code' => '1220', 'name' => ['en' => 'Employee advances', 'ar' => 'سلف وعهد العاملين'], 'control' => true, 'monetary' => true, 'role' => 'employee_advances'],
            ['code' => '1230', 'name' => ['en' => 'Advances to suppliers', 'ar' => 'دفعات مقدمة للموردين'], 'control' => true, 'role' => 'supplier_advances'],
            ['code' => '1240', 'name' => ['en' => 'Loans granted', 'ar' => 'قروض ممنوحة للغير'], 'monetary' => true, 'role' => 'loans_receivable'],
            ['code' => '1250', 'name' => ['en' => 'Due from group companies', 'ar' => 'مستحق من شركات المجموعة'], 'monetary' => true, 'role' => 'intercompany_receivable'],
            ['code' => '1290', 'name' => ['en' => 'Allowance for doubtful accounts', 'ar' => 'مخصص ديون مشكوك في تحصيلها'], 'contra' => true, 'monetary' => true, 'role' => 'doubtful_accounts_allowance'],
        ]],
        ['code' => '1300', 'name' => ['en' => 'Inventory', 'ar' => 'المخزون'], 'children' => [
            ['code' => '1301', 'name' => ['en' => 'Merchandise', 'ar' => 'بضاعة'], 'role' => 'inventory'],
            ['code' => '1310', 'name' => ['en' => 'Raw materials', 'ar' => 'خامات'], 'role' => 'raw_materials'],
            ['code' => '1320', 'name' => ['en' => 'Work in progress', 'ar' => 'إنتاج تحت التشغيل'], 'role' => 'work_in_progress'],
            ['code' => '1330', 'name' => ['en' => 'Finished goods', 'ar' => 'إنتاج تام'], 'role' => 'finished_goods'],
            ['code' => '1340', 'name' => ['en' => 'Packaging and supplies', 'ar' => 'مواد تعبئة ومهمات'], 'role' => 'supplies'],
        ]],
        ['code' => '1400', 'name' => ['en' => 'Other current assets', 'ar' => 'أصول متداولة أخرى'], 'children' => [
            ['code' => '1401', 'name' => ['en' => 'Prepaid expenses', 'ar' => 'مصروفات مدفوعة مقدما'], 'role' => 'prepaid_expenses'],
            ['code' => '1410', 'name' => ['en' => 'Input VAT', 'ar' => 'ضريبة القيمة المضافة على المشتريات'], 'monetary' => true, 'role' => 'vat_input'],
            ['code' => '1420', 'name' => ['en' => 'Withholding tax receivable', 'ar' => 'ضريبة خصم من المنبع مدينة'], 'monetary' => true, 'role' => 'withholding_receivable'],
            ['code' => '1430', 'name' => ['en' => 'Accrued revenue', 'ar' => 'إيرادات مستحقة'], 'monetary' => true, 'role' => 'accrued_revenue'],
        ]],
        ['code' => '1500', 'name' => ['en' => 'Fixed assets', 'ar' => 'الأصول الثابتة'], 'children' => [
            ['code' => '1501', 'name' => ['en' => 'Fixed assets at cost', 'ar' => 'الأصول الثابتة بالتكلفة'], 'role' => 'fixed_assets'],
            ['code' => '1580', 'name' => ['en' => 'Asset disposals in progress', 'ar' => 'أصول تحت الاستبعاد'], 'role' => 'asset_disposals'],
            ['code' => '1590', 'name' => ['en' => 'Accumulated depreciation', 'ar' => 'مجمع الإهلاك'], 'contra' => true, 'role' => 'accumulated_depreciation'],
        ]],
        ['code' => '1700', 'name' => ['en' => 'Investments', 'ar' => 'الاستثمارات'], 'children' => [
            ['code' => '1701', 'name' => ['en' => 'Investments in subsidiaries', 'ar' => 'استثمارات في شركات تابعة'], 'role' => 'investments_in_subsidiaries'],
            ['code' => '1801', 'name' => ['en' => 'Goodwill', 'ar' => 'الشهرة'], 'role' => 'goodwill'],
        ]],
    ]],
    ['code' => '2000', 'name' => ['en' => 'Liabilities', 'ar' => 'الالتزامات'], 'type' => 'liability', 'children' => [
        ['code' => '2100', 'name' => ['en' => 'Payables', 'ar' => 'الدائنون'], 'children' => [
            ['code' => '2101', 'name' => ['en' => 'Accounts payable', 'ar' => 'الموردون'], 'control' => true, 'monetary' => true, 'role' => 'accounts_payable'],
            ['code' => '2110', 'name' => ['en' => 'Post-dated cheques issued', 'ar' => 'شيكات مؤجلة الدفع'], 'monetary' => true, 'role' => 'notes_payable'],
            ['code' => '2120', 'name' => ['en' => 'Advances from customers', 'ar' => 'دفعات مقدمة من العملاء'], 'control' => true, 'role' => 'customer_advances'],
            ['code' => '2130', 'name' => ['en' => 'Accrued expenses', 'ar' => 'مصروفات مستحقة'], 'monetary' => true, 'role' => 'accrued_expenses'],
            ['code' => '2140', 'name' => ['en' => 'Salaries payable', 'ar' => 'رواتب مستحقة'], 'monetary' => true, 'role' => 'salaries_payable'],
            ['code' => '2150', 'name' => ['en' => 'Deferred revenue', 'ar' => 'إيرادات مؤجلة'], 'role' => 'deferred_revenue'],
            ['code' => '2160', 'name' => ['en' => 'Goods received, not invoiced', 'ar' => 'بضاعة مستلمة لم تصل فواتيرها'], 'role' => 'goods_received'],
            ['code' => '2170', 'name' => ['en' => 'Due to group companies', 'ar' => 'مستحق لشركات المجموعة'], 'monetary' => true, 'role' => 'intercompany_payable'],
        ]],
        ['code' => '2200', 'name' => ['en' => 'Taxes and contributions', 'ar' => 'الضرائب والاشتراكات'], 'children' => [
            ['code' => '2201', 'name' => ['en' => 'Output VAT', 'ar' => 'ضريبة القيمة المضافة على المبيعات'], 'monetary' => true, 'role' => 'vat_output'],
            ['code' => '2210', 'name' => ['en' => 'Withholding tax payable', 'ar' => 'ضريبة خصم من المنبع دائنة'], 'monetary' => true, 'role' => 'withholding_payable'],
            ['code' => '2220', 'name' => ['en' => 'Payroll tax payable', 'ar' => 'ضريبة كسب العمل'], 'monetary' => true, 'role' => 'payroll_tax_payable'],
            ['code' => '2230', 'name' => ['en' => 'Social insurance payable', 'ar' => 'التأمينات الاجتماعية'], 'monetary' => true, 'role' => 'social_insurance_payable'],
            ['code' => '2240', 'name' => ['en' => 'Income tax payable', 'ar' => 'ضريبة الدخل المستحقة'], 'monetary' => true, 'role' => 'income_tax_payable'],
        ]],
        ['code' => '2300', 'name' => ['en' => 'Loans', 'ar' => 'القروض'], 'children' => [
            ['code' => '2301', 'name' => ['en' => 'Bank loans', 'ar' => 'قروض بنكية'], 'monetary' => true, 'role' => 'loans_payable'],
        ]],
        ['code' => '2400', 'name' => ['en' => 'Provisions', 'ar' => 'المخصصات'], 'children' => [
            ['code' => '2401', 'name' => ['en' => 'Provision for claims', 'ar' => 'مخصص مطالبات'], 'role' => 'provisions'],
        ]],
    ]],
    ['code' => '3000', 'name' => ['en' => 'Equity', 'ar' => 'حقوق الملكية'], 'type' => 'equity', 'children' => [
        ['code' => '3101', 'name' => ['en' => 'Capital', 'ar' => 'رأس المال'], 'role' => 'capital'],
        ['code' => '3110', 'name' => ['en' => 'Legal reserve', 'ar' => 'الاحتياطي القانوني'], 'role' => 'legal_reserve'],
        ['code' => '3201', 'name' => ['en' => 'Retained earnings', 'ar' => 'الأرباح المرحلة'], 'role' => 'retained_earnings'],
        ['code' => '3301', 'name' => ['en' => 'Owner current account', 'ar' => 'جاري الشركاء'], 'role' => 'owner_current'],
        ['code' => '3401', 'name' => ['en' => 'Currency translation reserve', 'ar' => 'احتياطي ترجمة العملات'], 'role' => 'translation_reserve'],
        ['code' => '3501', 'name' => ['en' => 'Revaluation surplus', 'ar' => 'فائض إعادة التقييم'], 'role' => 'revaluation_surplus'],
        ['code' => '3601', 'name' => ['en' => 'Non-controlling interests', 'ar' => 'حقوق الحصص غير المسيطرة'], 'role' => 'non_controlling_interests'],
        ['code' => '3901', 'name' => ['en' => 'Opening balance equity', 'ar' => 'أرصدة افتتاحية وسيطة'], 'role' => 'opening_balances'],
    ]],
    ['code' => '4000', 'name' => ['en' => 'Revenue', 'ar' => 'الإيرادات'], 'type' => 'revenue', 'children' => [
        ['code' => '4101', 'name' => ['en' => 'Sales', 'ar' => 'المبيعات'], 'role' => 'sales_revenue'],
        ['code' => '4102', 'name' => ['en' => 'Services', 'ar' => 'إيرادات خدمات'], 'role' => 'service_revenue'],
        ['code' => '4103', 'name' => ['en' => 'Sales to group companies', 'ar' => 'مبيعات لشركات المجموعة'], 'role' => 'intercompany_revenue'],
        ['code' => '4190', 'name' => ['en' => 'Sales returns', 'ar' => 'مردودات المبيعات'], 'contra' => true, 'role' => 'sales_returns'],
        ['code' => '4191', 'name' => ['en' => 'Sales discounts', 'ar' => 'خصم مسموح به'], 'contra' => true, 'role' => 'sales_discounts'],
        ['code' => '4201', 'name' => ['en' => 'Other income', 'ar' => 'إيرادات أخرى'], 'role' => 'other_income'],
        ['code' => '4202', 'name' => ['en' => 'Gains on disposal of assets', 'ar' => 'أرباح استبعاد أصول'], 'role' => 'asset_disposal_gain'],
        ['code' => '4210', 'name' => ['en' => 'Interest income', 'ar' => 'فوائد دائنة'], 'role' => 'interest_income'],
        ['code' => '4220', 'name' => ['en' => 'Dividend income', 'ar' => 'إيرادات توزيعات أرباح'], 'role' => 'dividend_income'],
        ['code' => '4301', 'name' => ['en' => 'Realized exchange gains', 'ar' => 'أرباح فروق عملة محققة'], 'role' => 'fx_gain_realized'],
        ['code' => '4302', 'name' => ['en' => 'Unrealized exchange gains', 'ar' => 'أرباح فروق عملة غير محققة'], 'role' => 'fx_gain_unrealized'],
    ]],
    ['code' => '5000', 'name' => ['en' => 'Expenses', 'ar' => 'المصروفات'], 'type' => 'expense', 'children' => [
        ['code' => '5100', 'name' => ['en' => 'Cost of sales', 'ar' => 'تكلفة المبيعات'], 'children' => [
            ['code' => '5101', 'name' => ['en' => 'Cost of goods sold', 'ar' => 'تكلفة البضاعة المباعة'], 'role' => 'cost_of_goods_sold'],
            ['code' => '5102', 'name' => ['en' => 'Purchases from group companies', 'ar' => 'مشتريات من شركات المجموعة'], 'role' => 'intercompany_expenses'],
            ['code' => '5110', 'name' => ['en' => 'Production variances', 'ar' => 'انحرافات الإنتاج'], 'role' => 'production_variances'],
            ['code' => '5120', 'name' => ['en' => 'Manufacturing overhead', 'ar' => 'تكاليف صناعية غير مباشرة'], 'role' => 'manufacturing_overhead'],
            ['code' => '5130', 'name' => ['en' => 'Inventory differences', 'ar' => 'فروق الجرد'], 'role' => 'inventory_differences'],
        ]],
        ['code' => '5200', 'name' => ['en' => 'Operating expenses', 'ar' => 'المصروفات التشغيلية'], 'children' => [
            ['code' => '5201', 'name' => ['en' => 'Salaries and wages', 'ar' => 'رواتب وأجور'], 'role' => 'salaries_expense'],
            ['code' => '5202', 'name' => ['en' => 'Social insurance, employer share', 'ar' => 'حصة الشركة في التأمينات الاجتماعية'], 'role' => 'social_insurance_expense'],
            ['code' => '5210', 'name' => ['en' => 'Rent', 'ar' => 'إيجارات'], 'role' => 'rent_expense'],
            ['code' => '5220', 'name' => ['en' => 'Utilities', 'ar' => 'كهرباء ومياه وغاز'], 'role' => 'utilities_expense'],
            ['code' => '5230', 'name' => ['en' => 'Freight', 'ar' => 'مصاريف نقل'], 'role' => 'freight_expense'],
            ['code' => '5240', 'name' => ['en' => 'Marketing', 'ar' => 'تسويق وإعلان'], 'role' => 'marketing_expense'],
            ['code' => '5250', 'name' => ['en' => 'General expenses', 'ar' => 'مصروفات عمومية'], 'role' => 'general_expense'],
            ['code' => '5260', 'name' => ['en' => 'Depreciation', 'ar' => 'إهلاك'], 'role' => 'depreciation_expense'],
            ['code' => '5270', 'name' => ['en' => 'Bad debts', 'ar' => 'ديون معدومة'], 'role' => 'bad_debt_expense'],
            ['code' => '5280', 'name' => ['en' => 'Stamp duty', 'ar' => 'ضريبة الدمغة'], 'role' => 'stamp_duty_expense'],
            ['code' => '5290', 'name' => ['en' => 'Losses on disposal of assets', 'ar' => 'خسائر استبعاد أصول'], 'role' => 'asset_disposal_loss'],
            ['code' => '5291', 'name' => ['en' => 'Impairment of assets', 'ar' => 'خسائر اضمحلال أصول'], 'role' => 'impairment_loss'],
        ]],
        ['code' => '5300', 'name' => ['en' => 'Finance costs', 'ar' => 'المصروفات التمويلية'], 'children' => [
            ['code' => '5301', 'name' => ['en' => 'Bank charges', 'ar' => 'مصاريف بنكية'], 'role' => 'bank_charges'],
            ['code' => '5302', 'name' => ['en' => 'Interest', 'ar' => 'فوائد'], 'role' => 'interest_expense'],
            ['code' => '5310', 'name' => ['en' => 'Realized exchange losses', 'ar' => 'خسائر فروق عملة محققة'], 'role' => 'fx_loss_realized'],
            ['code' => '5311', 'name' => ['en' => 'Unrealized exchange losses', 'ar' => 'خسائر فروق عملة غير محققة'], 'role' => 'fx_loss_unrealized'],
            ['code' => '5320', 'name' => ['en' => 'Rounding differences', 'ar' => 'فروق تقريب'], 'role' => 'fx_rounding'],
        ]],
        ['code' => '5400', 'name' => ['en' => 'Income tax', 'ar' => 'ضريبة الدخل'], 'children' => [
            ['code' => '5401', 'name' => ['en' => 'Income tax expense', 'ar' => 'مصروف ضريبة الدخل'], 'role' => 'income_tax_expense'],
        ]],
    ]],
];
