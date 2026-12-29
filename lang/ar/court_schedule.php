<?php

return [
    'title' => 'جدول الملاعب',
    'navigation' => 'جدول الملاعب',
    'previous' => 'اليوم السابق',
    'next' => 'اليوم التالي',
    'time' => 'الوقت',
    'free' => 'متاح',
    'blocked' => 'مغلق',
    'paid' => 'مدفوع',
    'balance' => 'المتبقي',
    'empty' => 'لا توجد ساعات للملاعب في هذا اليوم.',
    'today' => 'اليوم',
    'now' => 'الآن',
    'awaiting_payment' => 'بانتظار الدفع',
    'summary' => [
        'booked' => 'المحجوز',
        'hours' => 'ساعة',
        'occupancy' => 'نسبة الإشغال',
        'paid' => 'المدفوع حتى الآن',
        'to_collect' => 'المتبقي للتحصيل في الملعب',
    ],
    'actions' => [
        'block' => 'إغلاق وقت',
        'unblock' => 'فتح وقت',
        'book_hour' => 'احجز هذه الساعة',
        'block_hour' => 'أغلق هذه الساعة',
        'unblock_hour' => 'افتح هذه الساعة',
    ],
    'fields' => [
        'court' => 'الملعب',
        'date' => 'اليوم',
        'from' => 'من',
        'to' => 'إلى',
        'to_helper' => 'وقت قبل "من" يعني بعد منتصف الليل.',
    ],
    'notify' => [
        'blocked' => 'تم إغلاق :count ساعة',
        'unblocked' => 'تم فتح :count ساعة',
        'skipped' => 'لم تتغير لأنها محجوزة: :times',
    ],
];
