-- Urdu name of a dish (30 Dec 2026). For the record only: api.php adds this column by
-- itself the first time a dish is saved in Admin > Menu Items. Safe to run by hand, once
-- or again. It adds one empty column and changes no existing data.
ALTER TABLE menu_items ADD COLUMN IF NOT EXISTS name_urdu VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL;
