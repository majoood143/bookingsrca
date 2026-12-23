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
    'actions' => [
        'block' => 'إغلاق وقت',
        'unblock' => 'فتح وقت',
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
