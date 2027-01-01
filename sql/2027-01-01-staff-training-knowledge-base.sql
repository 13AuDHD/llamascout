CREATE TABLE IF NOT EXISTS staff_training_topics (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(180) NOT NULL UNIQUE, description VARCHAR(500) NOT NULL DEFAULT '',
 sort_order INT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS staff_training_articles (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 topic_id INT UNSIGNED NOT NULL, seed_key VARCHAR(100) NULL UNIQUE,
 title VARCHAR(180) NOT NULL, summary VARCHAR(500) NOT NULL DEFAULT '', content MEDIUMTEXT NOT NULL,
 status ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
 created_by BIGINT UNSIGNED NULL, updated_by BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 INDEX staff_training_article_topic (topic_id,status,title),
 CONSTRAINT staff_training_article_topic_fk FOREIGN KEY (topic_id) REFERENCES staff_training_topics(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS staff_training_revisions (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 article_id INT UNSIGNED NOT NULL, editor_id BIGINT UNSIGNED NULL,
 snapshot_json MEDIUMTEXT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX staff_training_revision_article (article_id,id),
 CONSTRAINT staff_training_revision_article_fk FOREIGN KEY (article_id) REFERENCES staff_training_articles(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS staff_training_images (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, article_id INT UNSIGNED NOT NULL,
 mime VARCHAR(32) NOT NULL, image_data MEDIUMBLOB NOT NULL,
 alt_text VARCHAR(255) NOT NULL, caption VARCHAR(500) NOT NULL DEFAULT '',
 created_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX staff_training_image_article (article_id,id),
 CONSTRAINT staff_training_image_article_fk FOREIGN KEY (article_id) REFERENCES staff_training_articles(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
