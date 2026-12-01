<?php

/**
 * Lao text of the gift envelope Excel and PDF exports (decided 2026-11-30: both files are
 * entirely in Lao). Wording follows the frontend's lo.json, so the files read like the app.
 */
return [
    'gift_envelopes' => [
        'sheet' => 'ຊອງຂອງຂວັນ',
        'title' => 'ຊອງຂອງຂວັນ',
        'meta' => 'ສົ່ງອອກວັນທີ :date · ຈຳນວນເງິນເປັນ :currency',
        'total' => 'ລວມ :count ຊອງທີ່ນັບ',
        'drafts_not_counted' => ' (:count ສະບັບຮ່າງ ບໍ່ໄດ້ນັບ)',
        'headers' => [
            'number' => 'ລຳດັບ',
            'full_name' => 'ຊື່ ແລະ ນາມສະກຸນ',
            'guest_group' => 'ກຸ່ມແຂກ',
            'side' => 'ຝ່າຍ',
            'received_date' => 'ໄດ້ຮັບວັນທີ',
            'amount' => 'ຈຳນວນເງິນ (:currency)',
            'notes' => 'ລາຍລະອຽດ',
            'draft' => 'ສະບັບຮ່າງ',
        ],
        'draft' => [
            'yes' => 'ແມ່ນ',
            'no' => 'ບໍ່',
        ],
    ],

    'side' => [
        'groom' => 'ຝ່າຍເຈົ້າບ່າວ',
        'bride' => 'ຝ່າຍເຈົ້າສາວ',
        'none' => 'ບໍ່ໄດ້ລະບຸຝ່າຍ',
    ],

    /*
     * Default guest groups are stored in English (GuestGroup::DEFAULT_NAMES) and shown in Lao
     * while unrenamed, like the frontend's guestGroup keys. A renamed or custom group is
     * exported exactly as typed.
     */
    'guest_groups' => [
        "Groom's family" => 'ຄອບຄົວເຈົ້າບ່າວ',
        "Bride's family" => 'ຄອບຄົວເຈົ້າສາວ',
        'Relatives' => 'ຍາດພີ່ນ້ອງ',
        'Friends' => 'ໝູ່ເພື່ອນ',
        'Colleagues' => 'ເພື່ອນຮ່ວມງານ',
        'Neighbors' => 'ເພື່ອນບ້ານ',
        'Other' => 'ອື່ນໆ',
    ],
];
