<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Centralized WhatsApp Message Templates (Bangla)
    |--------------------------------------------------------------------------
    | Placeholders:
    | {customer_name}, {customer_code}, {invoice_no}, {items}, {delivery_date},
    | {grand_total}, {paid}, {total_paid}, {due}, {ready_due_line},
    | {invoice_link}, {tracking_link}, {polish_link}, {note},
    | {company_phone}, {company_name}
    */

    'invoice' => "আসসালামু আলাইকুম, *{customer_name}*\n\nআপনার অর্ডারটি কনফার্ম হয়েছে ✅\n\n🧾 ইনভয়েস: *{invoice_no}*\n🪑 পণ্য: {items}\n📅 সম্ভাব্য ডেলিভারি: {delivery_date}\n\n💰 মোট বিল: {grand_total}\n✔️ জমা: {paid}\n⏳ বাকি: *{due}*\n\n📄 আপনার ইনভয়েস:\n{invoice_link}\n\n📍 আপনার অর্ডার এখন কোন অবস্থায় আছে, যেকোনো সময় এই লিংকে দেখুন:\n{tracking_link}\n\nযেকোনো প্রয়োজনে: {company_phone}\nধন্যবাদ,\n*{company_name}*",

    'ready_to_deliver' => "আসসালামু আলাইকুম, *{customer_name}*\n\nসুখবর! আপনার অর্ডার *{invoice_no}* ডেলিভারির জন্য প্রস্তুত 🎉\n\n🪑 {items}\n{ready_due_line}\n\nডেলিভারির সময় ঠিক করতে কল করুন: {company_phone}\n\n📄 আপনার ইনভয়েস:\n{invoice_link}\n\n📍 আপনার অর্ডার এখন কোন অবস্থায় আছে, যেকোনো সময় এই লিংকে দেখুন:\n{tracking_link}\n\nধন্যবাদ,\n*{company_name}*",

    'all_paid_invoice' => "আসসালামু আলাইকুম, *{customer_name}*\n\nআপনার অর্ডার *{invoice_no}* সফলভাবে ডেলিভারি হয়েছে এবং সম্পূর্ণ পেমেন্ট পরিশোধিত ✅\n\n💰 মোট পরিশোধ: {total_paid}\n\n📄 আপনার ALL PAID ইনভয়েস:\n{invoice_link}\n\n📍 অর্ডারের সম্পূর্ণ বিবরণ যেকোনো সময় দেখুন:\n{tracking_link}\n\nসার্ভিসের প্রয়োজনে যোগাযোগ করুন: {company_phone}\nআমাদের উপর আস্থা রাখার জন্য অসংখ্য ধন্যবাদ 🙏\n\n*{company_name}*",

    'revised_invoice' => "আসসালামু আলাইকুম, *{customer_name}*\n\nআপনার অর্ডার *{invoice_no}* আপডেট করা হয়েছে 📝\n\n💰 নতুন মোট বিল: {grand_total}\n✔️ জমা: {paid}\n⏳ বাকি: *{due}*\n\n📄 আপনার আপডেট ইনভয়েস:\n{invoice_link}\n\n📍 আপনার অর্ডার এখন কোন অবস্থায় আছে, যেকোনো সময় এই লিংকে দেখুন:\n{tracking_link}\n\nযেকোনো প্রয়োজনে: {company_phone}\nধন্যবাদ,\n*{company_name}*",

    'polish_confirmation' => "আসসালামু আলাইকুম, *{customer_name}*\n\nআপনার ফার্নিচারের পলিশ শেষ পর্যায়ে 🎨 ছবি দেখে ডিজাইন ও কালার কনফার্ম করুন\n\n🧾 ইনভয়েস: *{invoice_no}*\n🪑 পণ্য: {items}{note}\n\n📍 ছবি দেখে কনফার্ম করুন:\n{polish_link}\n\nযেকোনো প্রয়োজনে: {company_phone}\nধন্যবাদ,\n*{company_name}*",

    'servicing_opened' => "আসসালামু আলাইকুম, *{customer_name}*\n\nআপনার সার্ভিসিং অনুরোধ আমরা পেয়েছি 🛠️\n\n🧾 ইনভয়েস: *{invoice_no}*\n\n📍 সার্ভিসিং আপডেট যেকোনো সময় এই লিংকে দেখুন:\n{tracking_link}\n\nযেকোনো প্রয়োজনে: {company_phone}\nধন্যবাদ,\n*{company_name}*",

    'servicing_completed' => "আসসালামু আলাইকুম, *{customer_name}*\n\nআপনার সার্ভিসিং সম্পন্ন হয়েছে ✅\n\n🧾 ইনভয়েস: *{invoice_no}*\n\n📍 অর্ডারের বিস্তারিত যেকোনো সময় দেখুন:\n{tracking_link}\n\nযেকোনো প্রয়োজনে: {company_phone}\nধন্যবাদ,\n*{company_name}*",

    'order_cancelled' => "আসসালামু আলাইকুম, *{customer_name}*\n\nআপনার অর্ডার *{invoice_no}* বাতিল করা হয়েছে।\n\n📍 অর্ডারের বিস্তারিত দেখুন:\n{tracking_link}\n\nযেকোনো প্রয়োজনে: {company_phone}\nধন্যবাদ,\n*{company_name}*",

    'tracking_query' => 'আসসালামু আলাইকুম {company_name}, আমার অর্ডার {invoice_no} ({customer_code}) সম্পর্কে কিছু জানতে চাই।',

    'tracking_confirm' => 'আসসালামু আলাইকুম {company_name}, আমি আমার অর্ডার {invoice_no} এর পলিশ করা ছবিগুলো দেখেছি — ডিজাইন ও ফিনিশ ঠিক আছে, ডেলিভারির জন্য কনফার্ম করলাম।',
];
