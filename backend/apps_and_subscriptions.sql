-- Run ONCE, as a MySQL user that may CREATE tables and GRANT (the web user 'bluesky_app' can't):
--   sudo mysql bluesky < apps_and_subscriptions.sql
-- Safe to run again: every statement is idempotent.
--
-- One person can use several Blue Sky apps, so which apps a customer may open is kept in two tables:
--   apps               the catalog: one row per app (app_id is the same number as customers.app_code)
--   app_subscriptions  one row per customer per app, with its status and dates
-- Each app asks 'is this customer's subscription Active?' when it is opened (bsved: sign-in and start-up;
-- Blue Sky Video Editor mobile: before it accepts an upload). Managing a subscription is a one-row change:
--   sudo php /var/www/html/scripts/app_subscriptions.php set someone@example.com 1003 Suspended "reason"
-- Until this file has been run, the apps keep working and simply don't check subscriptions.

CREATE TABLE IF NOT EXISTS apps (
  app_id       INT          NOT NULL PRIMARY KEY,           -- = customers.app_code
  app_name     VARCHAR(100) NOT NULL,
  description  VARCHAR(500) NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY apps_name_uq (app_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_subscriptions (
  subscription_id   INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
  customer_id       INT          NOT NULL,                   -- customers.id (the customer's row for this app)
  app_id            INT          NOT NULL,                   -- apps.app_id
  status            ENUM('Active','Unsubscribed','Suspended') NOT NULL DEFAULT 'Active',
  subscribed_at     DATETIME     NOT NULL,
  unsubscribed_at   DATETIME     NULL,                       -- set while status = 'Unsubscribed'
  suspended_at      DATETIME     NULL,                       -- set while status = 'Suspended'
  status_changed_at DATETIME     NOT NULL,
  last_opened_at    DATETIME     NULL,                       -- last time the customer opened the app
  plan              VARCHAR(50)  NULL,                       -- room for the planned paid tier
  notes             VARCHAR(255) NULL,                       -- why it was suspended, who asked to cancel, ...
  UNIQUE KEY subs_customer_app_uq (customer_id, app_id),
  KEY subs_app_status_idx (app_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO apps (app_id, app_name, description) VALUES
  (1001, 'Blue Sky Post',                       'Blue Sky Post'),
  (1002, 'Blue Sky Video Editor (mobile)',      'Phone app that sends clips to datacommlab.com, where Claude plans the edit and FFmpeg renders it.'),
  (1003, 'Blue Sky Video Editor (desktop)',     'Installable Windows editor (bsved): edits locally with FFmpeg; registered users only.');

-- Everyone already registered keeps access: one Active subscription per existing customer row.
INSERT IGNORE INTO app_subscriptions (customer_id, app_id, status, subscribed_at, status_changed_at, notes)
SELECT c.id, c.app_code, 'Active', NOW(), NOW(), 'existing customer when subscriptions were introduced'
FROM customers c JOIN apps a ON a.app_id = c.app_code;

-- The web app's DB user may read and update both (never delete subscriptions: keep the history).
GRANT SELECT, INSERT, UPDATE ON bluesky.apps              TO 'bluesky_app'@'localhost';
GRANT SELECT, INSERT, UPDATE ON bluesky.app_subscriptions TO 'bluesky_app'@'localhost';
