<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | The following language lines contain the default error messages used by
    | the validator class. Some of these rules have multiple versions such
    | as the size rules. Feel free to modify each of these messages.
    |
    */

    'accepted'             => 'يجب قبول :attribute.',
    'active_url'           => ':attribute ليس رابطًا صالحًا.',
    'after'                => ':attribute يجب أن يكون بعد :date.',
    'after_or_equal'       => ':attribute يجب أن يكون في :date أو بعده.',
    'alpha'                => ':attribute يجب أن يحتوي على حروف فقط.',
    'alpha_dash'           => ':attribute يجب أن يحتوي على حروف وأرقام وشرطات فقط.',
    'alpha_num'            => ':attribute يجب أن يحتوي على حروف وأرقام فقط.',
    'array'                => ':attribute يجب أن يكون قائمة.',
    'before'               => ':attribute يجب أن يكون قبل :date.',
    'before_or_equal'      => ':attribute يجب أن يكون في :date أو قبله.',
    'between'              => [
        'numeric' => ':attribute يجب أن يكون بين :min و :max.',
        'file'    => ':attribute يجب أن يكون حجمه بين :min و :max كيلو بايت.',
        'string'  => ':attribute يجب أن يكون طوله بين :min و :max حرفًا.',
        'array'   => ':attribute يجب أن يحتوي على بين :min و :max عنصر.',
    ],
    'boolean'              => 'قيمة :attribute غير صحيحة.',
    'confirmed'            => ':attribute غير متطابق مع التأكيد.',
    'date'                 => ':attribute ليس تاريخًا صالحًا.',
    'date_equals'          => ':attribute يجب أن يكون مساويًا لـ :date.',
    'date_format'          => ':attribute لا يطابق التنسيق :format.',
    'different'            => ':attribute و :other يجب أن يكونا مختلفين.',
    'digits'               => ':attribute يجب أن يكون :digits رقمًا.',
    'digits_between'       => ':attribute يجب أن يكون بين :min و :max رقمًا.',
    'dimensions'           => ':attribute أبعاد الصورة غير صالحة.',
    'distinct'             => ':attribute يحتوي على قيمة مكررة.',
    'email'                => ':attribute يجب أن يكون بريدًا إلكترونيًا صالحًا.',
    'ends_with'            => ':attribute يجب أن ينتهي بأحد: :values.',
    'enum'                 => ':attribute غير مسمى.',
    'exists'               => ':attribute المختار غير موجود.',
    'expires_at'           => ':attribute يجب أن يكون تاريخًا مستقبليًا.',
    'filled'               => ':attribute مطلوب.',
    'gt'                   => [
        'numeric' => ':attribute يجب أن يكون أكبر من :value.',
        'file'    => ':attribute يجب أن يكون حجمه أكبر من :value كيلو بايت.',
        'string'  => ':attribute يجب أن يكون طوله أكبر من :value حرفًا.',
        'array'   => ':attribute يجب أن يحتوي على أكثر من :value عنصر.',
    ],
    'gte'                  => [
        'numeric' => ':attribute يجب أن يكون أكبر من أو مساويًا لـ :value.',
        'file'    => ':attribute يجب أن يكون حجمه أكبر من أو مساويًا لـ :value كيلو بايت.',
        'string'  => ':attribute يجب أن يكون طوله أكبر من أو مساويًا لـ :value حرفًا.',
        'array'   => ':attribute يجب أن يحتوي على :value عنصر أو أكثر.',
    ],
    'image'                => ':attribute يجب أن تكون صورة.',
    'in'                   => ':attribute غير محدد.',
    'in_array'             => ':attribute غير موجود في :other.',
    'integer'              => ':attribute يجب أن يكون رقمًا صحيحًا.',
    'ip'                   => ':attribute يجب أن يكون عنوان IP صالحًا.',
    'ipv4'                 => ':attribute يجب أن يكون عنوان IPv4 صالحًا.',
    'ipv6'                 => ':attribute يجب أن يكون عنوان IPv6 صالحًا.',
    'json'                 => ':attribute يجب أن يكون نص JSON صالحًا.',
    'lt'                   => [
        'numeric' => ':attribute يجب أن يكون أصغر من :value.',
        'file'    => ':attribute يجب أن يكون حجمه أصغر من :value كيلو بايت.',
        'string'  => ':attribute يجب أن يكون طوله أصغر من :value حرفًا.',
        'array'   => ':attribute يجب أن يحتوي على أقل من :value عنصر.',
    ],
    'lte'                  => [
        'numeric' => ':attribute يجب أن يكون أصغر من أو مساويًا لـ :value.',
        'file'    => ':attribute يجب أن يكون حجمه أصغر من أو مساويًا لـ :value كيلو بايت.',
        'string'  => ':attribute يجب أن يكون طوله أصغر من أو مساويًا لـ :value حرفًا.',
        'array'   => ':attribute يجب أن يحتوي على :value عنصر أو أقل.',
    ],
    'max'                  => [
        'numeric' => ':attribute يجب ألا يزيد عن :max.',
        'file'    => ':attribute يجب ألا يزيد حجمه عن :max كيلو بايت.',
        'string'  => ':attribute يجب ألا يزيد طوله عن :max حرفًا.',
        'array'   => ':attribute يجب ألا يزيد عن :max عنصر.',
    ],
    'mimes'                => ':attribute يجب أن يكون ملفًا من نوع: :values.',
    'mimetypes'            => ':attribute يجب أن يكون ملفًا من نوع: :values.',
    'min'                  => [
        'numeric' => ':attribute يجب ألا يقل عن :min.',
        'file'    => ':attribute يجب ألا يقل حجمه عن :min كيلو بايت.',
        'string'  => ':attribute يجب ألا يقل طوله عن :min حرفًا.',
        'array'   => ':attribute يجب ألا يقل عن :min عنصر.',
    ],
    'not_in'               => ':attribute غير محدد.',
    'not_regex'            => ':attribute بصيغة غير صالحة.',
    'numeric'              => ':attribute يجب أن يكون رقمًا.',
    'present'              => ':attribute مطلوب.',
    'regex'                => ':attribute بصيغة غير صالحة.',
    'required'             => 'حقل :attribute مطلوب.',
    'required_if'          => 'حقل :attribute مطلوب عندما يكون :other هو :value.',
    'required_unless'      => 'حقل :attribute مطلوب إلا إذا كان :other هو :values.',
    'required_with'        => 'حقل :attribute مطلوب عند وجود :values.',
    'required_with_all'    => 'حقل :attribute مطلوب عند وجود :values.',
    'required_without'     => 'حقل :attribute مطلوب عند عدم وجود :values.',
    'required_without_all' => 'حقل :attribute مطلوب عند عدم وجود أي من :values.',
    'same'                 => ':attribute و :other يجب أن يكونا متطابقين.',
    'size'                 => [
        'numeric' => ':attribute يجب أن يكون مساويًا لـ :size.',
        'file'    => ':attribute يجب أن يكون حجمه :size كيلو بايت.',
        'string'  => ':attribute يجب أن يكون طوله :size حرفًا.',
        'array'   => ':attribute يجب أن يحتوي على :size عنصر.',
    ],
    'starts_with'          => ':attribute يجب أن يبدأ بأحد: :values.',
    'string'               => ':attribute يجب أن يكون نصًا.',
    'timezone'             => ':attribute يجب أن تكون منطقة زمنية صالحة.',
    'unique'               => ':attribute مستخدم بالفعل.',
    'uploaded'             => ':attribute فشل في الرفع.',
    'url'                  => 'صيغة :attribute غير صحيحة.',
    'uuid'                 => ':attribute يجب أن يكون معرّفًا فريدًا صالحًا (UUID).',

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Attributes
    |--------------------------------------------------------------------------
    |
    | The attribute names below are used when no custom attribute name is
    | supplied by the controller, so raw database column names are not shown.
    |
    */

    'attributes' => [
        'name' => 'الاسم',
        'phone' => 'الموبايل',
        'email' => 'البريد الإلكتروني',
        'password' => 'كلمة المرور',
        'code' => 'الكود',
        'amount' => 'المبلغ',
        'note' => 'الملاحظة',
        'reason' => 'السبب',
        'location_id' => 'الموقع',
        'item_id' => 'الصنف',
        'qty' => 'الكمية',
        'unit' => 'الوحدة',
        'category_id' => 'التصنيف',
        'supplier_id' => 'المورد',
        'user_id' => 'المستخدم',
        'role_id' => 'الدور',
        'status' => 'الحالة',
        'date' => 'التاريخ',
        'day' => 'اليوم',
        'at' => 'التاريخ والوقت',
        'address' => 'العنوان',
        'area' => 'المنطقة',
        'city' => 'المدينة',
        'delivery_fee' => 'رسوم التوصيل',
        'pay_method' => 'طريقة الدفع',
        'driver_id' => 'السائق',
        'ref' => 'المرجع',
        'method' => 'الطريقة',
        'opening_cash' => 'رصيد البداية',
        'counted_cash' => 'المعدود',
        'expected_cash' => 'المتوقع',
        'shift_id' => 'الوردية',
        'cashier' => 'الكاشير',
        'scale_plu' => 'PLU الميزان',
        'shelf_days' => 'مدة الصلاحية',
        'arm' => 'الذراع',
        'kind' => 'النوع',
        'family_id' => 'العائلة',
        'parent_id' => 'العائلة الأم',
        'tag' => 'الوسم',
        'barcodes' => 'الباركود',
        'active' => 'مفعل',
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Messages
    |--------------------------------------------------------------------------
    |
    | You may specify custom messages per attribute/rule.
    |
    */

    'custom' => [
        'phone' => [
            'regex' => 'رقم الموبايل غير صحيح (مثال: 0109998877).',
        ],
        'email' => [
            'email' => 'البريد الإلكتروني غير صالح.',
            'unique' => 'البريد الإلكتروني مستخدم بالفعل.',
        ],
        'code' => [
            'unique' => 'الكود مستخدم بالفعل.',
        ],
    ],

];
