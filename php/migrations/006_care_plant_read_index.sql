ALTER TABLE care_events
 ADD INDEX care_plant_archive(user_id,plant_id,type,deleted,source_valid,event_day,id,at_kind,occurred_at,source_at,soil_condition),
 DROP INDEX user_id_2;
