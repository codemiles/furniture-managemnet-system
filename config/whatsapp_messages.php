<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Centralized WhatsApp Message Templates (Bangla)
    |--------------------------------------------------------------------------
    | Placeholders:
    | {customer_name}, {customer_code}, {invoice_no}, {models},
    | {total}, {paid}, {due}, {note}, {link}, {company_name}
    */

    'invoice' => "আসসালামু আলাইকুম {customer_name},\nআপনার অর্ডার ({invoice_no}) কনফার্ম হয়েছে।\nমোট বিল: {total} টাকা\nজমা: {paid} টাকা\nবাকি (ডিউ): {due} টাকা\nইনভয়েস ও অর্ডার স্ট্যাটাস দেখতে লিংকে ক্লিক করুন:\n{link}\nধন্যবাদ — {company_name}",

    'revised_invoice' => "আসসালামু আলাইকুম {customer_name},\nআপনার অর্ডার ({invoice_no}) আপডেট করা হয়েছে।\nনতুন মোট বিল: {total} টাকা\nবাকি (ডিউ): {due} টাকা\nআপডেট ইনভয়েস দেখতে লিংকে ক্লিক করুন:\n{link}\nধন্যবাদ — {company_name}",

    'all_paid_invoice' => "আসসালামু আলাইকুম {customer_name},\nআপনার অর্ডার ({invoice_no}) সফলভাবে ডেলিভারি সম্পন্ন হয়েছে এবং সম্পূর্ণ পেমেন্ট পরিশোধ হয়েছে।\nআমাদের সাথে থাকার জন্য অসংখ্য ধন্যবাদ!\nALL PAID ইনভয়েস ডাউনলোড করুন:\n{link}\n— {company_name}",

    'polish_confirmation' => "আসসালামু আলাইকুম {customer_name},\nআপনার অর্ডার ({invoice_no}{models}) এর পলিশের কাজ সম্পন্ন হয়েছে।\nডেলিভারির আগে নিচের লিংক থেকে ছবিগুলো দেখে ডিজাইন ও ফিনিশ ঠিক আছে কিনা কনফার্ম করুন:{note}\n{link}\nধন্যবাদ — {company_name}",

    'ready_to_deliver' => "আসসালামু আলাইকুম {customer_name},\nআপনার অর্ডার ({invoice_no}) ডেলিভারির জন্য সম্পূর্ণ প্রস্তুত!\nডেলিভারির সময় বাকি (ডিউ): {due} টাকা\nবিস্তারিত দেখুন:\n{link}\nধন্যবাদ — {company_name}",

    'servicing_opened' => "আসসালামু আলাইকুম {customer_name},\nআপনার অর্ডার ({invoice_no}) এর সার্ভিসিং রিকোয়েস্ট আমরা পেয়েছি।\nআমাদের টিম দ্রুত সমাধানের কাজ শুরু করছে।\nআপডেট দেখতে:\n{link}\nধন্যবাদ — {company_name}",

    'servicing_completed' => "আসসালামু আলাইকুম {customer_name},\nআপনার অর্ডার ({invoice_no}) এর সার্ভিসিং কাজ সফলভাবে সম্পন্ন হয়েছে।\nকোনো প্রয়োজনে আমাদের সাথে যোগাযোগ করুন।\nবিস্তারিত:\n{link}\nধন্যবাদ — {company_name}",

    'order_cancelled' => "আসসালামু আলাইকুম {customer_name},\nআপনার অর্ডার ({invoice_no}) বাতিল করা হয়েছে।\nযেকোনো তথ্য বা নতুন অর্ডারের জন্য আমাদের সাথে যোগাযোগ করতে পারেন।\nধন্যবাদ — {company_name}",

    'tracking_query' => 'আসসালামু আলাইকুম {company_name}, আমার অর্ডার {invoice_no} ({customer_code}) সম্পর্কে কিছু জানতে চাই।',

    'tracking_confirm' => 'আসসালামু আলাইকুম {company_name}, আমি আমার অর্ডার {invoice_no} এর পলিশ করা ছবিগুলো দেখেছি — ডিজাইন ও ফিনিশ ঠিক আছে, ডেলিভারির জন্য কনফার্ম করলাম।',
];
