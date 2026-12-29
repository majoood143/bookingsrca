<?php

return [
    // Navigation
    'navigation_group' => 'إدارة الفعاليات',
    'navigation_label' => 'رموز الخصم',
    'singular'         => 'رمز خصم',
    'plural'           => 'رموز الخصم',

    // Form sections
    'section_details'  => 'تفاصيل الرمز',
    'section_discount' => 'الخصم',
    'section_validity' => 'الصلاحية',
    'section_scope'    => 'النطاق (الفعالية)',

    // Form fields
    'field_code'                 => 'الرمز',
    'field_name'                 => 'الاسم / التسمية',
    'field_description'          => 'الوصف',
    'field_discount_type'        => 'نوع الخصم',
    'field_discount_value_pct'   => 'نسبة الخصم (%)',
    'field_discount_value_fixed' => 'مبلغ الخصم',
    'field_valid_from'           => 'صالح من',
    'field_valid_until'          => 'صالح حتى',
    'field_max_uses'             => 'الحد الأقصى للاستخدام',
    'field_max_uses_helper'      => 'اتركه فارغاً للاستخدام غير المحدود.',
    'field_is_active'            => 'مفعّل',
    'field_event'                 => 'الفعالية (اختياري)',
    'field_event_helper'          => 'اتركه فارغاً للسماح باستخدام الرمز على جميع الفعاليات.',
    'field_restricted_mobile'          => 'لرقم هاتف محدد فقط',
    'field_restricted_mobile_helper'   => 'اختياري. يعمل الرمز عندها فقط إذا كان رقم هاتف الحجز هو هذا الرقم (قسائم الفائزين في الألعاب).',
    'field_max_discount_amount'        => 'الحد الأقصى للخصم',
    'field_max_discount_amount_helper' => 'حد أعلى اختياري للخصم بالنسبة المئوية، مثل 50% بحد أقصى 20 ر.ع.',

    // Discount types
    'type_percentage' => 'نسبة مئوية (%)',
    'type_fixed'      => 'مبلغ ثابت',

    // Table columns
    'col_code'        => 'الرمز',
    'col_name'        => 'الاسم',
    'col_discount'    => 'الخصم',
    'col_event'       => 'الفعالية',
    'col_used'        => 'الاستخدامات',
    'col_valid_until' => 'ينتهي',
    'col_active'      => 'مفعّل',

    // Filters
    'filter_active' => 'حالة التفعيل',
    'filter_type'   => 'نوع الخصم',
    'filter_event'  => 'الفعالية',

    // Values
    'all_events' => 'جميع الفعاليات',
    'no_expiry'  => 'بدون انتهاء',

    // Frontend labels
    'label'          => 'رمز الخصم',
    'placeholder'    => 'أدخل رمز الخصم',
    'apply'          => 'تطبيق',
    'applied'        => '✓ تم التطبيق',
    'remove'         => 'إزالة',
    'checking'       => 'جارٍ التحقق...',
    'discount_label' => 'خصم الكوبون',
    'subtotal_label' => 'المجموع الفرعي',
    'error'          => 'تعذّر التحقق من رمز الخصم. يرجى المحاولة مجدداً.',

    // Validation messages
    'invalid_code'      => 'رمز الخصم غير صحيح.',
    'code_inactive'     => 'رمز الخصم هذا غير مفعّل.',
    'code_not_started'  => 'رمز الخصم هذا لم يصبح صالحاً بعد.',
    'code_expired'      => 'انتهت صلاحية رمز الخصم هذا.',
    'code_used_up'      => 'وصل رمز الخصم هذا إلى الحد الأقصى للاستخدام.',
    'code_other_day' => 'رمز الخصم غير صالح لليوم الذي اخترته.',
    'code_restricted_mobile' => 'هذه القسيمة تعمل فقط برقم هاتف الفائز. أدخله كرقم هاتف الحاضر الأول.',
    'code_applied'      => 'تم تطبيق رمز الخصم! وفّرت :amount ريال عماني.',

    // Bookings relation manager
    'rel_bookings_title'       => 'الحجوزات التي استخدمت هذا الرمز',
    'rel_col_booking_reference' => 'رقم الحجز',
    'rel_col_customer'         => 'العميل',
    'rel_col_event'            => 'الفعالية',
    'rel_col_booking_date'     => 'تاريخ الحجز',
    'rel_col_discount'         => 'الخصم',
    'rel_col_total'            => 'الإجمالي',
    'rel_col_status'           => 'الحالة',
    'rel_col_payment_status'   => 'الدفع',
    'rel_col_created_at'       => 'تاريخ الإنشاء',
    'rel_export_bookings'      => 'تصدير الحجوزات',

    // Export
    'export_btn'            => 'تصدير CSV',
    'export_col_email'      => 'البريد الإلكتروني',
    'export_col_phone'      => 'الهاتف',
    'export_success_title'  => 'الملف جاهز',
    'export_success_body'   => 'تم إنشاء الملف :filename.',
    'export_download'       => 'تحميل',
];
