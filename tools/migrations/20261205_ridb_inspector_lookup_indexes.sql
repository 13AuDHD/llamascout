-- Run on the RIDB cache database, NOT the primary Llama Scout database.
-- Keep all cached source records; add only missing named lookup indexes.
CREATE INDEX IF NOT EXISTS ridb_inspect_feed_source ON ridb_raw_records (feed, source_record_id);
CREATE INDEX IF NOT EXISTS ridb_inspect_feed_entity ON ridb_raw_records (feed, entity_id);
CREATE INDEX IF NOT EXISTS ridb_inspect_feed_parent ON ridb_raw_records (feed, parent_id);
