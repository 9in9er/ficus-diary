ALTER TABLE care_events
 ADD COLUMN source_valid BOOLEAN GENERATED ALWAYS AS (
  CASE WHEN source_at REGEXP '^[1-9][0-9]{3}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])($|T([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9][.][0-9]{3}Z$)'
   THEN CAST(SUBSTRING(source_at,9,2) AS UNSIGNED)<=DAY(LAST_DAY(CONCAT(SUBSTRING(source_at,1,7),'-01')))
   ELSE FALSE END
 ) STORED,
 ADD COLUMN soil_condition VARCHAR(16) GENERATED ALWAYS AS (
  CASE WHEN type='soilCheck' AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.condition')) IN ('ready','slightlyMoist','wet') THEN JSON_UNQUOTE(JSON_EXTRACT(payload,'$.condition')) ELSE NULL END
 ) STORED,
 ADD INDEX care_owner_read(user_id,deleted,source_valid,type,event_day,plant_id,at_kind,occurred_at,source_at,soil_condition);
