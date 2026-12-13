-- Run ONCE, as a MySQL user that may ALTER the table (the web user 'bluesky_app' normally can't):
--   sudo mysql bluesky < customers_name_columns.sql
-- Adds the optional name parts used by Blue Sky Video Editor (bsve, mobile) and bsved (desktop).
-- The table is shared with Blue Sky Post: the new columns are nullable, so its rows and code are unaffected.
-- Running it twice fails harmlessly with "Duplicate column name".
--
--   middle_name  optional middle name or initial
--   suffix       optional: Sr., Jr., I, II, III ...
--   name_seq     NULL for the first customer with a given full name in an app; 1, 2, 3 ... (shown 01, 02, 03)
--                for later customers with the very same first + middle + last + suffix, so they can be told apart.
ALTER TABLE customers
  ADD COLUMN middle_name VARCHAR(50)       NULL AFTER first_name,
  ADD COLUMN suffix      VARCHAR(20)       NULL AFTER last_name,
  ADD COLUMN name_seq    SMALLINT UNSIGNED NULL AFTER suffix,
  ADD INDEX customers_fullname_idx (app_code, last_name, first_name);
