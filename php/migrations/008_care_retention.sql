-- Permanent minimal identity fences prevent resurrection with a different request key.
-- No event payload, capability or user text is retained here.
CREATE TABLE care_retired_events (
 user_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 plant_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 PRIMARY KEY(plant_id,id),
 FOREIGN KEY(user_id,plant_id) REFERENCES plants(user_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
