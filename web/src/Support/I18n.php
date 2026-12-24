<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Thai / English internationalization (i18n) helper for OPAC views & APIs.
 */
final class I18n
{
    public const DEFAULT_LOCALE = 'th';
    public const COOKIE_NAME = 'opac_lang';

    /** @var list<string> */
    public const SUPPORTED_LOCALES = ['th', 'en'];

    /**
     * Translation catalog keyed by locale ('th', 'en').
     *
     * @var array<string, array<string, string>>
     */
    private const STRINGS = [
        'th' => [
            // Navigation
            'nav.brand' => 'AI Library OPAC',
            'nav.search' => 'สืบค้น',
            'nav.resources' => 'ทรัพยากรและบริการ',
            'nav.course_reserves' => 'หนังสือสำรองรายวิชา',
            'nav.course_reserves_desc' => 'รายชื่อหนังสือประกอบการเรียนแต่ละวิชา',
            'nav.serials' => 'วารสารห้องสมุด',
            'nav.serials_desc' => 'วารสารวิชาการและฉบับล่าสุดในห้องสมุด',
            'nav.ai_librarian' => 'ผู้ช่วยบรรณารักษ์ AI',
            'nav.ai_librarian_desc' => 'ถาม-ตอบและค้นหาหนังสือด้วยภาษาธรรมชาติ',
            'nav.my_library' => 'ห้องสมุดของฉัน',
            'nav.member_dashboard' => 'แดชบอร์ดสมาชิก',
            'nav.group_circulation' => 'การยืมและการจอง',
            'nav.group_collections' => 'รายการและประวัติ',
            'nav.member_portal' => 'พอร์ทัลสมาชิก',
            'nav.my_lists' => 'รายการหนังสือของฉัน',
            'nav.reading_lists' => 'รายการอ่านของฉัน',
            'nav.holds' => 'รายการจองหนังสือ',
            'nav.checkouts' => 'รายการที่กำลังยืม',
            'nav.bookmarks' => 'หนังสือที่บันทึกไว้',
            'nav.history' => 'ประวัติการสืบค้น',
            'nav.interests' => 'หัวข้อที่สนใจ',
            'nav.admin' => 'ผู้ดูแลระบบ',
            'nav.admin_panel' => 'แผงควบคุมผู้ดูแลระบบ',
            'nav.admin_community' => 'ข่าวสารและรีวิวชุมชน',
            'nav.login' => 'เข้าสู่ระบบ',
            'nav.logout' => 'ออกจากระบบ',
            'nav.ai_assistant' => 'ผู้ช่วย AI',
            'nav.cart' => 'ตะกร้าหนังสือ',
            'nav.language' => 'ภาษา',
            'nav.lang_th' => 'ไทย',
            'nav.lang_en' => 'EN',
            'nav.theme_toggle' => 'สลับโหมดสว่าง/มืด',

            // Search Hero
            'hero.badge' => 'ระบบสืบค้นอัจฉริยะยุคใหม่',
            'hero.title' => 'สืบค้นหนังสือและทรัพยากรสารสนเทศ',
            'hero.subtitle' => 'ค้นหาด้วยภาษาธรรมชาติ คำสำคัญ ชื่อเรื่อง ผู้แต่ง ISBN หรือเลขเรียกหนังสือ พร้อมระบบแนะนำด้วย AI',
            'hero.search_placeholder' => 'พิมพ์ชื่อหนังสือ ผู้แต่ง หัวเรื่อง ISBN หรือคำถามที่ต้องการค้นหา...',
            'hero.search_btn' => 'ค้นหา',
            'hero.advanced_search' => 'ค้นหาขั้นสูง',
            'hero.catalog_count' => 'ทรัพยากรในฐานข้อมูล',

            // Filters & Sorting
            'filters.title' => 'ตัวกรองผลการสืบค้น',
            'filters.year_from' => 'ปีพิมพ์ตั้งแต่',
            'filters.year_to' => 'ถึงปีพิมพ์',
            'filters.language' => 'ภาษาของทรัพยากร',
            'filters.subject' => 'หัวเรื่อง',
            'filters.item_type' => 'ประเภททรัพยากร',
            'filters.branch' => 'ห้องสมุดสาขา',
            'filters.location' => 'ชั้นวาง / โซน',
            'filters.available_only' => 'เฉพาะหนังสือที่ว่างให้ยืม',
            'filters.sort' => 'เรียงลำดับตาม',
            'filters.sort_relevance' => 'ความเกี่ยวข้อง',
            'filters.sort_newest' => 'มาใหม่ล่าสุด',
            'filters.sort_year_desc' => 'ปีพิมพ์ (ใหม่ → เก่า)',
            'filters.sort_year_asc' => 'ปีพิมพ์ (เก่า → ใหม่)',
            'filters.sort_title_asc' => 'ชื่อเรื่อง (ก–ฮ / A–Z)',
            'filters.sort_rating_desc' => 'คะแนนรีวิวสูงสุด',
            'filters.apply' => 'ใช้ตัวกรอง',
            'filters.reset' => 'ล้างตัวกรอง',

            // Discovery Hub & Library News
            'discovery.title' => 'สำรวจทรัพยากรแนะนำ',
            'discovery.subtitle' => 'หนังสือมาใหม่ หนังสือยอดนิยม และข่าวประชาสัมพันธ์จากห้องสมุด',
            'discovery.new_arrivals' => 'หนังสือมาใหม่',
            'discovery.popular_books' => 'หนังสือยอดนิยม',
            'discovery.library_news' => 'ข่าวสารและกิจกรรมห้องสมุด',
            'discovery.view_all' => 'ดูทั้งหมด',
            'discovery.no_news' => 'ยังไม่มีข่าวสารประชาสัมพันธ์ในขณะนี้',
            'discovery.no_books' => 'ยังไม่มีรายการหนังสือแนะนำในขณะนี้',
            'discovery.pinned' => 'ปักหมุด',
            'discovery.cat_announcement' => 'ประกาศ',
            'discovery.cat_event' => 'กิจกรรม',
            'discovery.cat_new_service' => 'บริการใหม่',
            'discovery.cat_maintenance' => 'แจ้งปรับปรุงระบบ',

            // Book Detail
            'book.detail_title' => 'รายละเอียดทรัพยากรสารสนเทศ',
            'book.not_found' => 'ไม่พบรายการหนังสือที่ต้องการ',
            'book.author' => 'ผู้แต่ง',
            'book.publisher' => 'สำนักพิมพ์',
            'book.pub_year' => 'ปีที่พิมพ์',
            'book.isbn' => 'ISBN',
            'book.call_number' => 'เลขเรียกหนังสือ',
            'book.edition' => 'ครั้งที่พิมพ์',
            'book.language' => 'ภาษา',
            'book.subjects' => 'หัวเรื่อง',
            'book.abstract' => 'สาระสังเขป',
            'book.availability' => 'สถานะการยืม-คืน',
            'book.available' => 'ว่างให้ยืม',
            'book.checked_out' => 'ถูกยืมทั้งหมด',
            'book.place_hold' => 'จองหนังสือ',
            'book.bookmark' => 'บันทึกไว้',
            'book.add_to_list' => 'เพิ่มลงรายการ',
            'book.add_to_cart' => 'เพิ่มลงตะกร้า',
            'book.cite' => 'อ้างอิงบรรณานุกรม',
            'book.shelf_browse' => 'เดินดูหนังสือบนชั้นเดียวกัน',
            'book.serials' => 'ฉบับวารสารที่มีให้บริการ',
            'book.similar_books' => 'หนังสือที่คล้ายกัน',
            'book.back_to_search' => 'กลับไปหน้าสืบค้น',

            // MARC 21 Record View
            'marc.button' => 'MARC 21',
            'marc.title' => 'ข้อมูลบรรณานุกรม MARC 21',
            'marc.subtitle' => 'แสดงแท็ก ตัวบ่งชี้ และฟิลด์ย่อยทั้งหมดของระเบียนบรรณานุกรม',
            'marc.tab_tagged' => 'ตาราง MARC 21',
            'marc.tab_plain' => 'รูปแบบ MARC ข้อความ',
            'marc.tab_json' => 'Raw JSON',
            'marc.filter_placeholder' => 'กรองตาม Tag (เช่น 245, 650, 856) หรือข้อความ...',
            'marc.col_tag' => 'Tag',
            'marc.col_field' => 'ชื่อฟิลด์ (Field)',
            'marc.col_ind' => 'Ind',
            'marc.col_data' => 'ข้อมูล / Subfields',
            'marc.leader' => 'Leader (ข้อมูลนำระเบียน)',
            'marc.copy_plain' => 'คัดลอก MARC',
            'marc.copy_json' => 'คัดลอก JSON',
            'marc.copied' => 'คัดลอกแล้ว',
            'marc.no_data' => 'ไม่พบข้อมูล MARC 21 สำหรับรายการนี้',
            'marc.no_matches' => 'ไม่พบฟิลด์ MARC ที่ตรงกับคำค้นหา',
            'marc.fields_count' => 'ฟิลด์',

            // Shelf Map / Floor Guide
            'shelf_map.title' => 'แผนผังชั้นวางหนังสือ (Shelf Map)',
            'shelf_map.subtitle' => 'ตำแหน่งโซนและชั้นที่จัดเก็บหนังสือเล่มนี้ภายในห้องสมุด',
            'shelf_map.floor' => 'ชั้น',
            'shelf_map.zone' => 'โซนจัดเก็บ',
            'shelf_map.location' => 'ตำแหน่งชั้นวาง',
            'shelf_map.call_number' => 'เลขเรียกหนังสือ',
            'shelf_map.not_mapped' => 'ไม่พบข้อมูลโซนชั้นวางสำหรับเลขเรียกหนังสือนี้ กรุณาสอบถามบรรณารักษ์',
            'shelf_map.legend' => 'สัญลักษณ์แผนผัง',
            'shelf_map.floor_guide' => 'ผังแนะนำแต่ละชั้น',
            'shelf_map.you_are_here' => 'ตำแหน่งหนังสือเล่มนี้',

            // Reader Reviews & Moderation
            'reviews.title' => 'รีวิวจากผู้อ่าน',
            'reviews.write_review' => 'เขียนรีวิวหนังสือเล่มนี้',
            'reviews.your_rating' => 'ให้คะแนนหนังสือ',
            'reviews.review_placeholder' => 'แบ่งปันความคิดเห็นหรือสรุปเนื้อหาที่เป็นประโยชน์ต่อผู้อ่านท่านอื่น...',
            'reviews.submit' => 'ส่งรีวิว',
            'reviews.update' => 'แก้ไขรีวิว',
            'reviews.pending_notice' => 'รีวิวของคุณถูกส่งเรียบร้อยแล้ว และอยู่ระหว่างรอผู้ดูแลระบบตรวจสอบก่อนเผยแพร่',
            'reviews.pending_badge' => 'รอตรวจสอบ',
            'reviews.approved_badge' => 'อนุมัติแล้ว',
            'reviews.rejected_badge' => 'ไม่อนุมัติ',
            'reviews.no_reviews' => 'ยังไม่มีรีวิวสำหรับหนังสือเล่มนี้ เป็นคนแรกที่เขียนรีวิวเลย!',
            'reviews.login_to_review' => 'เข้าสู่ระบบเพื่อเขียนรีวิวและให้คะแนนหนังสือเล่มนี้',
            'reviews.avg_rating' => 'คะแนนเฉลี่ย',
            'reviews.review_count' => 'รีวิว',
            'reviews.moderation_title' => 'กลั่นกรองรีวิวผู้อ่าน',
            'reviews.approve' => 'อนุมัติ',
            'reviews.reject' => 'ปฏิเสธ',

            // User Tags
            'tags.title' => 'แท็กจากผู้อ่าน',
            'tags.add_placeholder' => 'เพิ่มแท็ก เช่น AI, เตรียมสอบ, หนังสือแนะนำ...',
            'tags.add_btn' => 'เพิ่มแท็ก',
            'tags.no_tags' => 'ยังไม่มีแท็กสำหรับหนังสือเล่มนี้',
            'tags.login_to_tag' => 'เข้าสู่ระบบเพื่อเพิ่มแท็กให้หนังสือเล่มนี้',
            'tags.remove_tag' => 'ลบแท็กของฉัน',
            'tags.your_tag' => 'แท็กที่คุณเพิ่ม',

            // Book Cart
            'cart.title' => 'ตะกร้าหนังสือ',
            'cart.empty' => 'ยังไม่มีหนังสือในตะกร้า',
            'cart.clear' => 'ล้างตะกร้า',
            'cart.export_citations' => 'ส่งออกบรรณานุกรม',
            'cart.items_count' => 'รายการในตะกร้า',
            'cart.added' => 'เพิ่มลงตะกร้าแล้ว',
            'cart.removed' => 'นำออกจากตะกร้าแล้ว',

            // Reading Lists
            'lists.title' => 'รายการหนังสือของฉัน',
            'lists.create_new' => 'สร้างรายการใหม่',
            'lists.public_list' => 'สาธารณะ',
            'lists.private_list' => 'ส่วนตัว',
            'lists.share_link' => 'ลิงก์สำหรับแชร์',
            'lists.copy_link' => 'คัดลอกลิงก์',
            'lists.empty' => 'ยังไม่มีรายการหนังสือ',

            // Admin Community & News
            'admin.community_title' => 'จัดการข่าวสารห้องสมุดและรีวิวชุมชน',
            'admin.news_management' => 'จัดการข่าวสารและประกาศ',
            'admin.review_moderation' => 'ตรวจสอบและอนุมัติรีวิวผู้อ่าน',
            'admin.create_news' => 'สร้างข่าวใหม่',
            'admin.edit_news' => 'แก้ไขข่าว',
            'admin.delete_news' => 'ลบข่าว',
            'admin.publish' => 'เผยแพร่',
            'admin.draft' => 'ฉบับร่าง',
            'admin.pinned' => 'ปักหมุดด้านบน',

            // Common Buttons & Messages
            'common.save' => 'บันทึก',
            'common.cancel' => 'ยกเลิก',
            'common.delete' => 'ลบ',
            'common.edit' => 'แก้ไข',
            'common.close' => 'ปิด',
            'common.loading' => 'กำลังโหลด...',
            'common.error' => 'เกิดข้อผิดพลาด กรุณาลองใหม่อีกครั้ง',
            'common.success' => 'ดำเนินการสำเร็จ',
            'common.confirm' => 'ยืนยัน',
            'common.search' => 'ค้นหา',
            'common.back' => 'ย้อนกลับ',
            'common.next' => 'ถัดไป',
            'common.prev' => 'ก่อนหน้า',
            'common.all' => 'ทั้งหมด',
        ],
        'en' => [
            // Navigation
            'nav.brand' => 'AI Library OPAC',
            'nav.search' => 'Search',
            'nav.resources' => 'Resources & Services',
            'nav.course_reserves' => 'Course Reserves',
            'nav.course_reserves_desc' => 'Required & recommended course readings',
            'nav.serials' => 'Library Serials',
            'nav.serials_desc' => 'Academic journals & latest issues',
            'nav.ai_librarian' => 'AI Librarian Assistant',
            'nav.ai_librarian_desc' => 'Ask questions & discover books naturally',
            'nav.my_library' => 'My Library',
            'nav.member_dashboard' => 'Member Dashboard',
            'nav.group_circulation' => 'Loans & Holds',
            'nav.group_collections' => 'Lists & History',
            'nav.member_portal' => 'Member Portal',
            'nav.my_lists' => 'My Lists',
            'nav.reading_lists' => 'My Reading Lists',
            'nav.holds' => 'My Holds',
            'nav.checkouts' => 'Current Checkouts',
            'nav.bookmarks' => 'Saved Books',
            'nav.history' => 'Search History',
            'nav.interests' => 'Interests',
            'nav.admin' => 'Admin',
            'nav.admin_panel' => 'Admin Dashboard',
            'nav.admin_community' => 'Community & News',
            'nav.login' => 'Sign In',
            'nav.logout' => 'Sign Out',
            'nav.ai_assistant' => 'AI Assistant',
            'nav.cart' => 'Book Cart',
            'nav.language' => 'Language',
            'nav.lang_th' => 'ไทย',
            'nav.lang_en' => 'EN',
            'nav.theme_toggle' => 'Toggle light/dark mode',

            // Search Hero
            'hero.badge' => 'Next-Gen Smart Library Discovery',
            'hero.title' => 'Search Books & Academic Resources',
            'hero.subtitle' => 'Search naturally by title, author, subject, ISBN, or call number with AI-powered recommendations.',
            'hero.search_placeholder' => 'Search by title, author, subject, ISBN, or ask a question...',
            'hero.search_btn' => 'Search',
            'hero.advanced_search' => 'Advanced Search',
            'hero.catalog_count' => 'Catalog Records',

            // Filters & Sorting
            'filters.title' => 'Refine Results',
            'filters.year_from' => 'Year From',
            'filters.year_to' => 'Year To',
            'filters.language' => 'Language',
            'filters.subject' => 'Subject',
            'filters.item_type' => 'Item Type',
            'filters.branch' => 'Library Branch',
            'filters.location' => 'Shelf / Location',
            'filters.available_only' => 'Available copies only',
            'filters.sort' => 'Sort By',
            'filters.sort_relevance' => 'Relevance',
            'filters.sort_newest' => 'Newest Arrivals',
            'filters.sort_year_desc' => 'Year (Newest First)',
            'filters.sort_year_asc' => 'Year (Oldest First)',
            'filters.sort_title_asc' => 'Title (A–Z)',
            'filters.sort_rating_desc' => 'Highest Rated',
            'filters.apply' => 'Apply Filters',
            'filters.reset' => 'Reset',

            // Discovery Hub & Library News
            'discovery.title' => 'Discovery Hub',
            'discovery.subtitle' => 'Explore new arrivals, popular reads, and the latest library news.',
            'discovery.new_arrivals' => 'New Arrivals',
            'discovery.popular_books' => 'Popular Books',
            'discovery.library_news' => 'Library News & Events',
            'discovery.view_all' => 'View All',
            'discovery.no_news' => 'No library announcements at this time.',
            'discovery.no_books' => 'No featured books available yet.',
            'discovery.pinned' => 'Pinned',
            'discovery.cat_announcement' => 'Announcement',
            'discovery.cat_event' => 'Event',
            'discovery.cat_new_service' => 'New Service',
            'discovery.cat_maintenance' => 'Maintenance',

            // Book Detail
            'book.detail_title' => 'Resource Details',
            'book.not_found' => 'Book record not found',
            'book.author' => 'Author',
            'book.publisher' => 'Publisher',
            'book.pub_year' => 'Publication Year',
            'book.isbn' => 'ISBN',
            'book.call_number' => 'Call Number',
            'book.edition' => 'Edition',
            'book.language' => 'Language',
            'book.subjects' => 'Subjects',
            'book.abstract' => 'Abstract',
            'book.availability' => 'Availability',
            'book.available' => 'Available',
            'book.checked_out' => 'All Checked Out',
            'book.place_hold' => 'Place Hold',
            'book.bookmark' => 'Bookmark',
            'book.add_to_list' => 'Add to List',
            'book.add_to_cart' => 'Add to Cart',
            'book.cite' => 'Cite',
            'book.shelf_browse' => 'Virtual Shelf Browse',
            'book.serials' => 'Serial Holdings',
            'book.similar_books' => 'Similar Books',
            'book.back_to_search' => 'Back to Search',

            // MARC 21 Record View
            'marc.button' => 'MARC 21',
            'marc.title' => 'MARC 21 Record View',
            'marc.subtitle' => 'All MARC 21 tags, indicators, and subfields for this bibliographic record',
            'marc.tab_tagged' => 'MARC 21 Tagged View',
            'marc.tab_plain' => 'Plain MARC',
            'marc.tab_json' => 'Raw JSON',
            'marc.filter_placeholder' => 'Filter by Tag (e.g. 245, 650, 856) or text...',
            'marc.col_tag' => 'Tag',
            'marc.col_field' => 'Field',
            'marc.col_ind' => 'Ind',
            'marc.col_data' => 'Data / Subfields',
            'marc.leader' => 'Leader',
            'marc.copy_plain' => 'Copy MARC',
            'marc.copy_json' => 'Copy JSON',
            'marc.copied' => 'Copied',
            'marc.no_data' => 'No MARC 21 record data available for this item.',
            'marc.no_matches' => 'No MARC fields match your filter.',
            'marc.fields_count' => 'fields',

            // Shelf Map / Floor Guide
            'shelf_map.title' => 'Shelf Map & Floor Guide',
            'shelf_map.subtitle' => 'Locate this item on the library floor plan.',
            'shelf_map.floor' => 'Floor',
            'shelf_map.zone' => 'Zone',
            'shelf_map.location' => 'Shelving Location',
            'shelf_map.call_number' => 'Call Number',
            'shelf_map.not_mapped' => 'No exact shelf zone mapped for this call number. Please ask a librarian.',
            'shelf_map.legend' => 'Map Legend',
            'shelf_map.floor_guide' => 'Floor Directory',
            'shelf_map.you_are_here' => 'Item Location',

            // Reader Reviews & Moderation
            'reviews.title' => 'Reader Reviews',
            'reviews.write_review' => 'Write a Review',
            'reviews.your_rating' => 'Your Rating',
            'reviews.review_placeholder' => 'Share your thoughts or helpful notes for other readers...',
            'reviews.submit' => 'Submit Review',
            'reviews.update' => 'Update Review',
            'reviews.pending_notice' => 'Your review has been submitted and is awaiting moderator approval.',
            'reviews.pending_badge' => 'Pending Review',
            'reviews.approved_badge' => 'Approved',
            'reviews.rejected_badge' => 'Rejected',
            'reviews.no_reviews' => 'No reviews yet. Be the first to review this book!',
            'reviews.login_to_review' => 'Sign in to rate and review this book.',
            'reviews.avg_rating' => 'Average Rating',
            'reviews.review_count' => 'reviews',
            'reviews.moderation_title' => 'Review Moderation',
            'reviews.approve' => 'Approve',
            'reviews.reject' => 'Reject',

            // User Tags
            'tags.title' => 'Reader Tags',
            'tags.add_placeholder' => 'Add a tag e.g. AI, Exam Prep, Recommended...',
            'tags.add_btn' => 'Add Tag',
            'tags.no_tags' => 'No tags yet for this book.',
            'tags.login_to_tag' => 'Sign in to tag this book.',
            'tags.remove_tag' => 'Remove my tag',
            'tags.your_tag' => 'Your tag',

            // Book Cart
            'cart.title' => 'Book Cart',
            'cart.empty' => 'Your book cart is empty.',
            'cart.clear' => 'Clear Cart',
            'cart.export_citations' => 'Export Citations',
            'cart.items_count' => 'items in cart',
            'cart.added' => 'Added to cart',
            'cart.removed' => 'Removed from cart',

            // Reading Lists
            'lists.title' => 'My Reading Lists',
            'lists.create_new' => 'Create New List',
            'lists.public_list' => 'Public',
            'lists.private_list' => 'Private',
            'lists.share_link' => 'Share Link',
            'lists.copy_link' => 'Copy Link',
            'lists.empty' => 'No reading lists yet.',

            // Admin Community & News
            'admin.community_title' => 'Library News & Community Moderation',
            'admin.news_management' => 'Library News Management',
            'admin.review_moderation' => 'Reader Review Moderation',
            'admin.create_news' => 'Create News',
            'admin.edit_news' => 'Edit News',
            'admin.delete_news' => 'Delete News',
            'admin.publish' => 'Published',
            'admin.draft' => 'Draft',
            'admin.pinned' => 'Pinned to top',

            // Common Buttons & Messages
            'common.save' => 'Save',
            'common.cancel' => 'Cancel',
            'common.delete' => 'Delete',
            'common.edit' => 'Edit',
            'common.close' => 'Close',
            'common.loading' => 'Loading...',
            'common.error' => 'An error occurred. Please try again.',
            'common.success' => 'Action completed successfully.',
            'common.confirm' => 'Confirm',
            'common.search' => 'Search',
            'common.back' => 'Back',
            'common.next' => 'Next',
            'common.prev' => 'Previous',
            'common.all' => 'All',
        ],
    ];

    /**
     * Normalize a locale string to 'th' or 'en', or null if unsupported.
     */
    public static function normalizeLocale(?string $locale): ?string
    {
        if ($locale === null) {
            return null;
        }
        $normalized = strtolower(trim($locale));
        return in_array($normalized, self::SUPPORTED_LOCALES, true) ? $normalized : null;
    }

    /**
     * Detect active UI locale ('th' or 'en').
     * Checks query['lang'] first (only if strictly 'th' or 'en'), then cookies['opac_lang'], defaulting to 'th'.
     *
     * @param array<string, mixed>|null $query
     * @param array<string, mixed>|null $cookies
     */
    public static function detectLocale(?array $query = null, ?array $cookies = null): string
    {
        $querySource = $query ?? $_GET;
        $cookieSource = $cookies ?? $_COOKIE;

        if (isset($querySource['lang']) && is_string($querySource['lang'])) {
            $fromQuery = self::normalizeLocale($querySource['lang']);
            if ($fromQuery !== null) {
                return $fromQuery;
            }
        }

        if (isset($cookieSource[self::COOKIE_NAME]) && is_string($cookieSource[self::COOKIE_NAME])) {
            $fromCookie = self::normalizeLocale($cookieSource[self::COOKIE_NAME]);
            if ($fromCookie !== null) {
                return $fromCookie;
            }
        }

        return self::DEFAULT_LOCALE;
    }

    /**
     * Translate a dot-separated key for the given locale, falling back to 'th' then key name.
     */
    public static function t(string $key, string $locale = self::DEFAULT_LOCALE): string
    {
        $lang = self::normalizeLocale($locale) ?? self::DEFAULT_LOCALE;
        if (isset(self::STRINGS[$lang][$key])) {
            return self::STRINGS[$lang][$key];
        }
        if (isset(self::STRINGS[self::DEFAULT_LOCALE][$key])) {
            return self::STRINGS[self::DEFAULT_LOCALE][$key];
        }
        return $key;
    }

    /**
     * Return all UI strings for the given locale for client-side JavaScript consumption.
     *
     * @return array<string, string>
     */
    public static function clientStrings(string $locale = self::DEFAULT_LOCALE): array
    {
        $lang = self::normalizeLocale($locale) ?? self::DEFAULT_LOCALE;
        return array_merge(self::STRINGS[self::DEFAULT_LOCALE], self::STRINGS[$lang] ?? []);
    }
}
