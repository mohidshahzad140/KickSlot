-- Dev-only demo bookings so the home page stats are not empty. Loaded after seed.sql by scripts/reset-dev-db.ps1.
-- One booking per court and day (first court of the sport at the arena) so the unique slot key never collides.
-- Hours stay between 17 and 22 so the peak window (17 to 23) applies to every hour.
INSERT INTO bookings (player_id, court_id, slot_date, hours, payment_mode, total_rs, pay_now_rs, due_at_ground_rs, status)
SELECT (SELECT id FROM users WHERE email = 'player2@kickslot.test'), c.id,
       CURDATE() + INTERVAL d.day_off DAY, d.hrs, 'online',
       COALESCE(c.peak_price, c.base_price) * (1 + LENGTH(d.hrs) - LENGTH(REPLACE(d.hrs, ',', ''))),
       COALESCE(c.peak_price, c.base_price) * (1 + LENGTH(d.hrs) - LENGTH(REPLACE(d.hrs, ',', ''))), 0, 'confirmed'
FROM (
  SELECT 1 AS arena_id, 'futsal' AS sport, 1 AS day_off, '19,20,21' AS hrs UNION ALL
  SELECT 1, 'futsal', 2, '20,21' UNION ALL
  SELECT 3, 'futsal', 1, '20,21,22' UNION ALL
  SELECT 3, 'futsal', 5, '19,20,21' UNION ALL
  SELECT 5, 'futsal', 3, '18,19' UNION ALL
  SELECT 7, 'padel', 1, '21,22' UNION ALL
  SELECT 7, 'padel', 3, '19,20' UNION ALL
  SELECT 9, 'padel', 2, '19,20,21' UNION ALL
  SELECT 10, 'padel', 4, '18,19' UNION ALL
  SELECT 14, 'padel', 6, '20,21' UNION ALL
  SELECT 18, 'cricket', 1, '19,20' UNION ALL
  SELECT 18, 'cricket', 4, '20,21,22' UNION ALL
  SELECT 20, 'cricket', 2, '18,19' UNION ALL
  SELECT 27, 'badminton', 1, '19,20' UNION ALL
  SELECT 27, 'table-tennis', 2, '20,21' UNION ALL
  SELECT 28, 'badminton', 3, '18,19,20' UNION ALL
  SELECT 33, 'snooker', 1, '21,22' UNION ALL
  SELECT 35, 'snooker', 2, '19,20,21' UNION ALL
  SELECT 36, 'snooker', 5, '20,21'
) d
JOIN courts c ON c.id = (SELECT MIN(c2.id) FROM courts c2 JOIN sports s ON s.id = c2.sport_id WHERE c2.arena_id = d.arena_id AND s.slug = d.sport);

INSERT INTO booking_slots (booking_id, court_id, slot_date, hour)
SELECT b.id, b.court_id, b.slot_date, n.h
FROM bookings b
JOIN (SELECT 17 AS h UNION ALL SELECT 18 UNION ALL SELECT 19 UNION ALL SELECT 20 UNION ALL SELECT 21 UNION ALL SELECT 22 UNION ALL SELECT 23) n
  ON FIND_IN_SET(n.h, b.hours) > 0
WHERE b.slot_date >= CURDATE() AND b.status = 'confirmed';

-- Two played games for the demo player that are not reviewed yet, so the review button can be shown.
-- Court 18 is the first padel court at arena 10 and court 37 the first cricket court at arena 18.
INSERT INTO bookings (player_id, court_id, slot_date, hours, payment_mode, total_rs, pay_now_rs, due_at_ground_rs, status) VALUES
 ((SELECT id FROM users WHERE email = 'player@kickslot.test'), 18, CURDATE() - INTERVAL 3 DAY, '19,20', 'online', 9000, 9000, 0, 'completed'),
 ((SELECT id FROM users WHERE email = 'player@kickslot.test'), 37, CURDATE() - INTERVAL 5 DAY, '20,21', 'online', 5000, 5000, 0, 'completed');

INSERT INTO booking_slots (booking_id, court_id, slot_date, hour)
SELECT b.id, b.court_id, b.slot_date, n.h
FROM bookings b
JOIN (SELECT 17 AS h UNION ALL SELECT 18 UNION ALL SELECT 19 UNION ALL SELECT 20 UNION ALL SELECT 21 UNION ALL SELECT 22) n
  ON FIND_IN_SET(n.h, b.hours) > 0
WHERE b.slot_date < CURDATE() AND b.status = 'completed';
