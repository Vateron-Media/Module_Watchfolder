-- watch module — version delta 1.4.0
-- Per-category TMDb/IMDb language selection, metadata source, multi-site subtitle downloads, and module settings.
ALTER TABLE `watch_folders`
    ADD COLUMN IF NOT EXISTS `metadata_source` varchar(32) COLLATE utf8_unicode_ci DEFAULT 'tmdb',
    ADD COLUMN IF NOT EXISTS `category_languages` text COLLATE utf8_unicode_ci DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `download_subtitles` tinyint(1) DEFAULT '0',
    ADD COLUMN IF NOT EXISTS `subtitle_languages` text COLLATE utf8_unicode_ci DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `subtitle_providers` text COLLATE utf8_unicode_ci DEFAULT NULL;
