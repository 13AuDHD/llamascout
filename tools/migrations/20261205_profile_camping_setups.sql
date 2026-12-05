-- Optional camping setup preferences are independent of historical visit answers.
ALTER TABLE community_profiles
    ADD COLUMN IF NOT EXISTS camping_setups LONGTEXT NULL;
